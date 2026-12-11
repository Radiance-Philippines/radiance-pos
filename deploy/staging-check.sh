#!/bin/bash
# Staging check (radiance-flow#16): is the staging copy up, on the release it should be, and safe?
#
#   POSV3_STAGING_PASSWORD='<the staging password>' deploy/staging-check.sh [<REL>]
#
# Checks, then one JSON summary on stdout (exit 1 when anything failed):
#   1. every shop's <check url>/<slug>/login answers 200 with X-Rpos-Release = REL (default: the release core/current names)
#   2. one sign-in with the staging password: GET the sign-in page (cookie jar, CSRF field), POST login/submit with it as
#      POSV3_STAGING_CHECK_USER (default: the first employee of the first shop who is not `super`); a redirect that is not
#      back to login, then the shop's home answers 200
#   3. run/flow.json and run/keys do not exist under the staging home (no Flow, no keys: nothing can go out)
# The test that the network is blocked is the unit's, outside.
#
# Environment (defaults in brackets): POSV3_STAGING_ROOT [/srv/data/staging/posv3]  RPOS_CHECK_URL [http://127.0.0.1:18400]
#   POSV3_STAGING_PASSWORD (required for check 2)  POSV3_STAGING_CHECK_USER  POSV3_SHOPS_FILE [/etc/posv3-staging/shops, else every tenants/ folder]
#   PHP [/usr/bin/php]
set -uo pipefail
ROOT=${POSV3_STAGING_ROOT:-/srv/data/staging/posv3}
RPOS_HOME=$ROOT/radiance-pos
BASE=${RPOS_CHECK_URL:-http://127.0.0.1:18400}
PHP=${PHP:-/usr/bin/php}
SHOPS_FILE=${POSV3_SHOPS_FILE:-/etc/posv3-staging/shops}
REL=${1:-$(basename "$(readlink "$RPOS_HOME/core/current" 2>/dev/null || echo none)")}

if [ -f "$SHOPS_FILE" ]; then
	mapfile -t shops < <(grep -vE '^\s*(#|$)' "$SHOPS_FILE" | tr -d ' \t')
else
	mapfile -t shops < <(find "$RPOS_HOME/tenants" -mindepth 1 -maxdepth 1 -type d -printf '%f\n' 2>/dev/null | sort)
fi
jars=$(mktemp -d)
trap 'rm -rf "$jars"' EXIT
lines=$(mktemp "$jars/lines.XXXXXX")
line() { printf '%s\t%s\t%s\t%s\n' "$1" "$2" "$3" "$4" >> "$lines"; } # check, subject, ok|fail, detail

# 1. every shop's sign-in page
for slug in "${shops[@]}"; do
	out=$(curl -s -o /dev/null -D - -w '\n%{http_code}' -L --max-redirs 5 -c "$jars/$slug" -b "$jars/$slug" --max-time 20 "$BASE/$slug/login" 2>/dev/null) || true
	code=$(printf '%s\n' "$out" | tail -n 1 | tr -dc '0-9'); [ -n "$code" ] || code=000
	rel=$(printf '%s\n' "$out" | tr -d '\r' | grep -i '^x-rpos-release:' | tail -n 1 | sed -E 's/^[^:]*:[[:space:]]*//; s/[[:space:]].*$//')
	if [ "$code" = 200 ] && [ "$rel" = "$REL" ]; then line login "$slug" ok "200 $rel"; else line login "$slug" fail "status $code, release ${rel:--}, wanted 200 $REL"; fi
done

# 2. one sign-in
password=${POSV3_STAGING_PASSWORD:-}
if [ -z "$password" ]; then
	line signin - fail "POSV3_STAGING_PASSWORD is not set"
elif [ ${#shops[@]} -eq 0 ]; then
	line signin - fail "no shops"
else
	slug=${shops[0]}
	user=${POSV3_STAGING_CHECK_USER:-$("$PHP" -r '$d = new PDO("sqlite:file:" . $argv[1] . "?mode=ro"); echo (string) $d->query("SELECT username FROM employees WHERE deleted = 0 AND lower(username) <> \"super\" AND hash_version = 2 ORDER BY person_id LIMIT 1")->fetchColumn();' "$RPOS_HOME/tenants/$slug/pos.sqlite" 2>/dev/null)}
	jar=$jars/signin
	page=$(curl -s -c "$jar" -b "$jar" --max-time 20 "$BASE/$slug/login")
	token=$(printf '%s' "$page" | grep -oE 'name="csrf_token"[^>]*value="[^"]+"|value="[^"]+"[^>]*name="csrf_token"' | head -n 1 | grep -oE 'value="[^"]+"' | cut -d'"' -f2)
	if [ -z "$user" ] || [ -z "$token" ]; then
		line signin "$slug" fail "no user ($user) or no CSRF field on the sign-in page"
	else
		# the password goes in on stdin (password@-), never in curl's arguments where ps would show it
		headers=$(printf '%s' "$password" | curl -s -o /dev/null -D - -c "$jar" -b "$jar" --max-time 20 --data-urlencode "csrf_token=$token" --data-urlencode "username=$user" --data-urlencode "password@-" "$BASE/$slug/login/submit")
		loc=$(printf '%s\n' "$headers" | tr -d '\r' | grep -i '^location:' | tail -n 1 | sed -E 's/^[^:]*:[[:space:]]*//')
		status=$(printf '%s\n' "$headers" | head -n 1 | tr -dc '0-9' | head -c 3)
		# the home may send an employee with no module on to another page: signed in is a 200 that is not the sign-in page
		home=$(curl -s -o /dev/null -L --max-redirs 5 -w '%{http_code} %{url_effective}' -c "$jar" -b "$jar" --max-time 20 "$BASE/$slug/")
		case $home in "200 "*/login*) home="sign-in page" ;; "200 "*) home=200 ;; esac
		case $loc in
			*login*|'') line signin "$slug" fail "status $status, redirected to '${loc:--}': the staging password was refused for $user" ;;
			*) if [ "$home" = 200 ]; then line signin "$slug" ok "$user signed in; home 200"; else line signin "$slug" fail "signed in but home answered $home"; fi ;;
		esac
	fi
fi

# 3. nothing that lets the shop talk to Flow or Radiance
for path in run/flow.json run/keys; do
	if [ -e "$RPOS_HOME/$path" ]; then line absent "$path" fail "exists"; else line absent "$path" ok "absent"; fi
done

"$PHP" -r '
	$checks = [];
	foreach (file($argv[1], FILE_IGNORE_NEW_LINES) as $l) {
		[$check, $subject, $state, $detail] = explode("\t", $l, 4);
		$checks[] = ["check" => $check, "subject" => $subject, "ok" => $state === "ok", "detail" => $detail];
	}
	$failed = count(array_filter($checks, static fn ($c) => !$c["ok"]));
	echo json_encode(["ok" => $failed === 0, "release" => $argv[2], "shops" => (int) $argv[3], "failed" => $failed, "checks" => $checks], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
	exit($failed === 0 ? 0 : 1);
' "$lines" "$REL" "${#shops[@]}"
