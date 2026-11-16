#!/bin/bash
# Radiance Flow, the real binary, against this repo's /_flow/run (#362). Runs on ribs02 inside the ribs-run copy:
#   ~/.claude/skills/ribs/scripts/ribs-run.sh posweb-flow -- 'FLOW_BIN=/srv/build/src/radiance-flow-bin/radiance-flow bash tests/flow/run-against-flow.sh'
# 1. radiance-flow serve with a temp flow.toml (tailnet = 127.0.0.1:<port>, compat off) and apps.toml (admin + posv3 tokens)
# 2. php -S 127.0.0.1:<port2> -t public (6 workers), RPOS_HOME = a temp home
# 3. Admin/PutHttpsRunner (name, url, queues ["posv3"]); its secret and the posv3 token go to run/flow.json
# 4. Jobs/Dispatch flow.selftest on queue posv3; 5. Jobs/Get until JOB_STATE_COMPLETED, check outputs and the log tail
# 6. a call signed by us with the lease Flow just used is refused; a bad signature, a wrong address and an unknown name too
# 7. both servers are killed by PID (also on error). Prints PASS lines and exits non-zero on the first failure.
set -uo pipefail
FLOW_BIN=${FLOW_BIN:-/srv/build/src/radiance-flow-bin/radiance-flow}
[ -x "$FLOW_BIN" ] || { echo "no $FLOW_BIN"; exit 2; }
ROOT=$(pwd)
WORK=$(mktemp -d "${TMPDIR:-/tmp}/flow-it.XXXXXX")
HOME_DIR=$WORK/home
mkdir -p "$HOME_DIR/run" "$WORK/data"
PIDS=()
cleanup() {
	for p in "${PIDS[@]}"; do kill "$p" 2>/dev/null; done
	for p in "${PIDS[@]}"; do wait "$p" 2>/dev/null; done
	rm -rf "$WORK"
}
trap cleanup EXIT
fail() { echo "FAIL: $*"; echo "--- flow log"; tail -30 "$WORK/flow.log" 2>/dev/null; echo "--- php log"; tail -30 "$WORK/php.log" 2>/dev/null; exit 1; }
pass() { echo "PASS: $*"; }

port() { php -r '$s = stream_socket_server("tcp://127.0.0.1:0"); echo parse_url(stream_socket_get_name($s, false), PHP_URL_PORT);'; }
P1=$(port); P2=$(port)

token_new() { # app scopes -> prints the token only
	"$FLOW_BIN" token new --app "$1" --name "$1-it" --scopes "$2" > "$WORK/token-$1.txt" || fail "token new $1"
	sed -n '/^  [0-9a-f]\{64\}$/p' "$WORK/token-$1.txt" | tr -d ' '
}
ADMIN=$(token_new admin admin)
POS=$(token_new posv3 'dispatch:posv3*,publish:pos.*,pipelines:posv3-*')
[ ${#ADMIN} -eq 64 ] && [ ${#POS} -eq 64 ] || fail "tokens"
{
	echo
	sed -n '/^\[\[token\]\]/,$p' "$WORK/token-admin.txt"
	echo
	sed -n '/^\[\[token\]\]/,$p' "$WORK/token-posv3.txt"
} > "$WORK/apps.toml"
cat > "$WORK/flow.toml" <<EOF
db = "$WORK/data/flow.sqlite"
apps = "$WORK/apps.toml"
tailnet = "127.0.0.1:$P1"
public_url = "http://127.0.0.1:$P1"
[compat]
enabled = false
[https_runner]
hold_every_s = 10
path = "/_flow/run"
EOF
chmod 600 "$WORK/flow.toml" "$WORK/apps.toml"

"$FLOW_BIN" serve --config "$WORK/flow.toml" > "$WORK/flow.log" 2>&1 &
PIDS+=($!)
PHP_CLI_SERVER_WORKERS=6 RPOS_HOME="$HOME_DIR" php -S "127.0.0.1:$P2" -t public > "$WORK/php.log" 2>&1 &
PIDS+=($!)

connect() { # token service method json -> body on stdout; the status goes to $WORK/code (a $(...) cannot set variables)
	curl -sS -m 20 -o "$WORK/body" -w '%{http_code}' -H "Authorization: Bearer $1" -H 'Content-Type: application/json' -H 'x-flow-actor: integration-test' \
		-d "$4" "http://127.0.0.1:$P1/radiance.flow.v1.$2/$3" > "$WORK/code" || return 1
	cat "$WORK/body"
}
http_code() { cat "$WORK/code"; }
for _ in $(seq 1 50); do
	curl -s -o /dev/null -m 1 "http://127.0.0.1:$P1/" && break
	sleep 0.2
done
for _ in $(seq 1 50); do
	curl -s -o /dev/null -m 1 "http://127.0.0.1:$P2/" && break
	sleep 0.2
done

# the site, before it has a flow.json: Flow is off, the address is 404
code=$(curl -s -o /dev/null -w '%{http_code}' -X POST "http://127.0.0.1:$P2/_flow/run")
[ "$code" = 404 ] || fail "no flow.json should answer 404, got $code"
pass "no run/flow.json: /_flow/run answers 404"

resp=$(connect "$ADMIN" Admin PutHttpsRunner "{\"name\":\"posv3-it\",\"url\":\"http://127.0.0.1:$P2\",\"queues\":[\"posv3\"]}") || fail "PutHttpsRunner"
[ "$(http_code)" = 200 ] || fail "PutHttpsRunner answered $(http_code): $resp"
SECRET=$(printf '%s' "$resp" | php -r '$d = json_decode(stream_get_contents(STDIN), true); echo $d["secret"] ?? "";')
[ ${#SECRET} -ge 16 ] || fail "no runner secret in $resp"
pass "registered the HTTPS runner"

php -r 'echo json_encode(["url" => $argv[1], "token" => $argv[2], "runner_secret" => $argv[3], "allow_ips" => ["127.0.0.1"]]);' "http://127.0.0.1:$P1" "$POS" "$SECRET" > "$HOME_DIR/run/flow.json"

resp=$(connect "$POS" Jobs Dispatch '{"spec":{"name":"flow.selftest","queue":"posv3","params":{"msg":"hello flow"},"timeoutS":60},"requestId":"it-1"}') || fail "Dispatch"
[ "$(http_code)" = 200 ] || fail "Dispatch answered $(http_code): $resp"
JOB=$(printf '%s' "$resp" | php -r '$d = json_decode(stream_get_contents(STDIN), true); echo $d["job"]["id"] ?? "";')
[ -n "$JOB" ] || fail "no job id in $resp"
pass "dispatched $JOB"

state=""
for _ in $(seq 1 60); do
	detail=$(connect "$POS" Jobs Get "{\"id\":\"$JOB\"}") || fail "Get"
	state=$(printf '%s' "$detail" | php -r '$d = json_decode(stream_get_contents(STDIN), true); echo $d["job"]["state"] ?? "";')
	case "$state" in JOB_STATE_COMPLETED) break ;; JOB_STATE_FAILED|JOB_STATE_CANCELLED) fail "job ended $state: $detail" ;; esac
	sleep 0.5
done
[ "$state" = JOB_STATE_COMPLETED ] || fail "job not completed (state '$state'): $detail"
printf '%s' "$detail" | php -r '
	$d = json_decode(stream_get_contents(STDIN), true);
	$out = $d["job"]["outputs"] ?? [];
	if (($out["echo"] ?? null) !== "hello flow") { fwrite(STDERR, "outputs: " . json_encode($out) . "\n"); exit(1); }
	$tail = base64_decode($d["attempts"][0]["outputTail"] ?? "");
	foreach (["selftest start", "selftest done"] as $want) {
		if (!str_contains($tail, $want)) { fwrite(STDERR, "log tail lacks \"$want\": $tail\n"); exit(1); }
	}
	// the checkpoint line is accepted by Flow (the run completed); a completed job keeps no checkpoint to read back
' || fail "outputs / log tail"
pass "completed: outputs {echo: hello flow}, log tail"

# a second call with the lease Flow used, signed by us, is refused (403); a bad signature (401), a stranger (404) too
LEASE=$(php -r '$l = json_decode(file_get_contents($argv[1]), true); echo end($l);' "$HOME_DIR/run/flow-leases.json")
[ -n "$LEASE" ] || fail "no lease was recorded in run/flow-leases.json"
signed() { # lease name params-json -> prints the status code; $BADSIG=1 breaks the signature
	php -r '
		[$_, $secret, $lease, $name, $params, $url, $bad] = $argv;
		$body = json_encode(["job" => ["id" => "X", "spec" => ["name" => $name, "params" => json_decode($params)]], "fence" => "1", "lease" => $lease, "attempt" => 1, "deadline" => (string) ((time() + 60) * 1000)]);
		$time = (string) time();
		$sig = "sha256=" . hash_hmac("sha256", "POST\n/_flow/run\n" . $time . "\n" . hash("sha256", $body), $secret);
		if ($bad === "1") { $sig = "sha256=" . str_repeat("0", 64); }
		$ch = curl_init($url);
		curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ["Content-Type: application/json", "X-Flow-Time: $time", "X-Flow-Signature: $sig"]]);
		curl_exec($ch);
		echo curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
	' "$SECRET" "$1" "$2" "$3" "http://127.0.0.1:$P2/_flow/run" "${BADSIG:-0}"
}
[ "$(signed "$LEASE" flow.selftest '{"msg":"again"}')" = 403 ] || fail "a reused lease should be 403"
pass "a reused lease is refused (403)"
[ "$(BADSIG=1 signed fresh-lease-1 flow.selftest '{}')" = 401 ] || fail "a bad signature should be 401"
pass "a bad signature is refused (401)"
[ "$(signed fresh-lease-2 rm.everything '{}')" = 404 ] || fail "an unknown handler should be 404"
pass "an unknown handler is 404"
[ "$(signed fresh-lease-3 flow.selftest '{"msg":"\u0007"}')" = 422 ] || fail "a bad parameter should be 422"
pass "a bad parameter is 422"
[ "$(signed fresh-lease-4 flow.selftest '{"msg":"ok"}')" = 200 ] || fail "a good signed call should be 200"
pass "a good signed call by us is 200 (and streams NDJSON)"

echo "ALL PASS"
