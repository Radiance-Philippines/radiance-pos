// FLOW_BIN=/path/to/radiance-flow node tools/live-ws-flow.mjs   (ribs02: /srv/build/src/radiance-flow-bin/radiance-flow-20249b0)
// The whole chain against a real, local Radiance Flow (radiance-flow#8, #15), nothing mocked but the browser page:
//   PHP: Radiance\LivePublish writes the shop's events -> Flow's Events/PublishBatch (core/Flow/Client)
//   PHP: Live_hub::ticket signs the screen's ticket with the shared secret
//   JS:  the vendored public/js/lib/flow-live.js (LiveLine) -> Flow's /ws, subscribe with that ticket -> the events,
//        only that person's, resumed from an offset after a reconnect.
// Flow runs as radiance-flow serve with [compat] (its secret file is the ticket key) and [ws] origins, as in
// radiance-flow contract/hub/run-flow.sh. Exits 0 when every check passed.
import { spawn, spawnSync } from 'node:child_process';
import { mkdtempSync, writeFileSync, readFileSync, rmSync, mkdirSync } from 'node:fs';
import { createHash, randomBytes } from 'node:crypto';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import vm from 'node:vm';
import assert from 'node:assert/strict';

const root = resolve(import.meta.dirname, '..');
const bin = process.env.FLOW_BIN;
if (!bin) { console.error('FLOW_BIN=<radiance-flow binary>'); process.exit(2); }
const port = Number(process.env.FLOW_PORT || 3913);
const dir = mkdtempSync(join(tmpdir(), 'live-ws-flow-'));
const secret = randomBytes(24).toString('hex');
const token = randomBytes(24).toString('hex');
const origin = 'https://posv3.example.test';
const sha = createHash('sha256').update(token).digest('hex');
writeFileSync(join(dir, 'live-secret'), secret, { mode: 0o600 });
writeFileSync(join(dir, 'apps.toml'), `[[token]]\napp = "posv3"\nname = "posv3"\nsha256 = "${sha}"\nscopes = ["publish:pos.*"]\n`);
writeFileSync(join(dir, 'flow.toml'), `db = "${dir}/flow.sqlite"\napps = "${dir}/apps.toml"\ntailnet = "127.0.0.1:${port}"\n[compat]\nsecret_file = "${dir}/live-secret"\norigins = ["${origin}"]\n[ws]\norigins = ["${origin}"]\n`);

// a shop home as the PHP side reads it: run/live-hub.json (the ticket's secret, publish_on_write) and run/flow.json
const home = join(dir, 'home');
mkdirSync(join(home, 'run'), { recursive: true });
mkdirSync(join(home, 'tenants/demo'), { recursive: true });
writeFileSync(join(home, 'run/live-hub.json'), JSON.stringify({ url: 'https://hub.example.test', secret, publish_on_write: true }));
writeFileSync(join(home, 'run/flow.json'), JSON.stringify({ url: `http://127.0.0.1:${port}`, token, runner_secret: 'r'.repeat(20), allow_ips: [] }));

const flow = spawn(bin, ['serve', '--config', join(dir, 'flow.toml')], { env: { ...process.env, RUST_LOG: 'warn' }, stdio: ['ignore', 'inherit', 'inherit'] });
const done = (code) => { flow.kill(); rmSync(dir, { recursive: true, force: true }); process.exit(code); };
process.on('uncaughtException', (e) => { console.error(e); done(1); });
process.on('unhandledRejection', (e) => { console.error(e); done(1); });

for (let i = 0; i < 100; i++) {
    try { if ((await fetch(`http://127.0.0.1:${port}/health`)).status === 200) break; } catch { /* not up yet */ }
    await new Promise((r) => setTimeout(r, 100));
}

// PHP: a shop file with events written through Events::emit in a transaction, published by LivePublish::flush
const php = `<?php
define('DB_PREFIX', ''); define('RPOS_TENANT', 'demo'); define('RPOS_TENANT_DIR', '${home}/tenants/demo');
require '${root}/core/autoload.php'; require '${root}/modules/db/Db.php'; require '${root}/modules/live/lib/Live_hub.php';
$file = '${home}/tenants/demo/pos.sqlite';
$db = Db::connect('default', ['driver' => 'sqlite', 'path' => $file, 'create' => true]);
$db->pdo()->exec('CREATE TABLE rpos_events (event_id INTEGER PRIMARY KEY AUTOINCREMENT, person_id INTEGER NOT NULL, type TEXT NOT NULL, payload TEXT NOT NULL, created_at TEXT NOT NULL)');
$db->pdo()->exec('CREATE TABLE app_config (k TEXT, v TEXT)');
$step = $argv[1];
if ($step === 'emit') {
    $db->transaction(function ($db) { Radiance\\Events::emit($db, [7, 8], 'notice', ['notice_id' => 1], '2026-11-17 08:00:00'); Radiance\\Events::emit($db, [7], 'chat', ['thread_id' => 2], '2026-11-17 08:00:01'); });
    echo json_encode(['sent' => Radiance\\LivePublish::flush()]);
}
`;
writeFileSync(join(dir, 'run.php'), php);
const runPhp = (step) => JSON.parse(spawnSync('php', [join(dir, 'run.php'), step], { encoding: 'utf8' }).stdout || '{}');
const ticket = spawnSync('php', ['-r', `require '${root}/modules/live/lib/Live_hub.php'; echo Live_hub::ticket('demo', 7, '${secret}');`], { encoding: 'utf8' }).stdout;
assert.ok(ticket.includes('.'), 'a ticket');
const wrong = spawnSync('php', ['-r', `require '${root}/modules/live/lib/Live_hub.php'; echo Live_hub::ticket('demo', 7, 'x' . '${secret}');`], { encoding: 'utf8' }).stdout;

// JS: the vendored client, in a vm that has the platform's WebSocket and TextDecoder (Flow checks Origin: set by the page)
class OriginWebSocket extends WebSocket { constructor(url) { super(url, { headers: { Origin: origin } }); } }
const lib = readFileSync(join(root, 'public/js/lib/flow-live.js'), 'utf8');
const sandbox = { WebSocket: OriginWebSocket, TextDecoder, TextEncoder, fetch, setTimeout, clearTimeout, setInterval, clearInterval, console, URL, crypto, BigInt, Uint8Array, ArrayBuffer, Date, Math, JSON, Promise, Error };
vm.createContext(sandbox);
vm.runInContext(lib + '\nthis.RadianceFlowLive = RadianceFlowLive;', sandbox);
const { connect } = sandbox.RadianceFlowLive;

const got = [];
const states = [];
const line = connect({ url: `ws://127.0.0.1:${port}/ws`, topic: 'pos.live', after: 0, ticket: async () => ticket, onEvent: (m) => got.push(m), onState: (s) => states.push(s) });
const until = async (ok, ms = 8000) => { const t = Date.now(); while (!ok()) { if (Date.now() - t > ms) { throw new Error('timeout: ' + JSON.stringify({ got, states })); } await new Promise((r) => setTimeout(r, 50)); } };
await until(() => states.includes('ws'));
console.log('ok  socket open and subscribed with the Live_hub ticket');

const first = runPhp('emit');
assert.equal(first.sent, 3, 'LivePublish sent the rows');
await until(() => got.length >= 2);
assert.deepEqual(got.map((m) => [m.id, m.type, m.data]), [[1, 'notice', { notice_id: 1 }], [3, 'chat', { thread_id: 2 }]], 'person 7 only (event 2 is person 8)');
console.log('ok  published on write, delivered to the person it is for, in order');

// reconnect resumes by offset: a second line that has seen offset 1 gets only what came after
const resumed = [];
const second = connect({ url: `ws://127.0.0.1:${port}/ws`, topic: 'pos.live', after: 1, ticket: async () => ticket, onEvent: (m) => resumed.push(m.id) });
await until(() => resumed.length >= 1);
assert.deepEqual(resumed, [3]);
console.log('ok  resume after offset 1 gave offset 3');
second.stop();

// a ticket signed with another secret is refused: no events, and the line keeps failing
const bad = [];
const badStates = [];
const refused = connect({ url: `ws://127.0.0.1:${port}/ws`, topic: 'pos.live', after: 0, ticket: async () => wrong, onEvent: (m) => bad.push(m), onState: (s) => badStates.push(s) });
await new Promise((r) => setTimeout(r, 1500));
refused.stop();
assert.deepEqual(bad, []);
assert.ok(!badStates.includes('ws'));
console.log('ok  a ticket with the wrong key is refused');

line.stop();
console.log('all checks passed');
done(0);
