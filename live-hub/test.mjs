// node --test live-hub/test.mjs: the hub's tickets (the same bytes posv3's Live_hub signs) and one real line end to
// end on a throwaway shop file: refused without a good ticket or from another site, the person's own events only,
// after the id the screen already has, then the next ones as they are written.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { mkdtempSync, mkdirSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { createHmac } from 'node:crypto';
import { DatabaseSync } from 'node:sqlite';

const SECRET = 'k'.repeat(40);
const dir = mkdtempSync(join(tmpdir(), 'live-hub-'));
process.env.LIVE_SECRET = SECRET;
process.env.TENANTS_DIR = dir;
process.env.ALLOWED_ORIGINS = 'https://posv3.radianceph.com';
process.env.LIVE_NO_LISTEN = '1';
const { verifyTicket, server } = await import('./server.mjs');

const b64 = (s) => Buffer.from(s).toString('base64').replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
const ticket = (shop, person, exp) => {
    const body = b64(JSON.stringify({ s: shop, p: person, e: exp }));
    return body + '.' + b64(createHmac('sha256', SECRET).update(body).digest());
};

test('a ticket from posv3 (modules/live/lib/Live_hub.php) is read the same', () => {
    // Live_hub::ticket('demo', 7, str_repeat('k', 40), 1700000000)
    const php = 'eyJzIjoiZGVtbyIsInAiOjcsImUiOjE3MDAwNDMyMDB9.o-OIYeomw59jP3S4rm88lcCify7-bW7xg0k4h14SC_o';
    assert.deepEqual(verifyTicket(php, SECRET, 1700000000), { shop: 'demo', person: 7 });
    assert.equal(verifyTicket(php, SECRET, 1700043201), null, 'expired');
    assert.equal(verifyTicket(php, 'x'.repeat(40), 1700000000), null, 'another secret');
    assert.equal(verifyTicket(php.replace('eyJzIjoiZGVtbyIs', 'eyJzIjoiZGVtbzIs'), SECRET, 1700000000), null, 'changed');
    assert.equal(verifyTicket(ticket('../etc', 1, 2e9), SECRET, 1700000000), null, 'not a shop name');
    assert.equal(verifyTicket(ticket('demo', 0, 2e9), SECRET, 1700000000), null, 'no person');
    assert.equal(verifyTicket('nonsense'), null);
});

test('a line: refused, then the person\'s own events in order', async () => {
    mkdirSync(join(dir, 'demo'));
    const db = new DatabaseSync(join(dir, 'demo', 'pos.sqlite'));
    db.exec('PRAGMA journal_mode = WAL');
    db.exec('CREATE TABLE rpos_events (event_id INTEGER PRIMARY KEY AUTOINCREMENT, person_id INTEGER NOT NULL, type TEXT NOT NULL, payload TEXT NOT NULL, created_at TEXT NOT NULL)');
    const add = db.prepare("INSERT INTO rpos_events (person_id, type, payload, created_at) VALUES (?, ?, ?, '2026-10-24 10:00:00')");
    add.run(7, 'notice', '{"notice_id":1}');
    add.run(8, 'chat', '{"secret":"not for 7"}');
    add.run(7, 'chat', '{"thread_id":3}');

    await new Promise((r) => server.listen(0, r));
    const port = server.address().port;
    const base = `http://127.0.0.1:${port}`;
    const good = ticket('demo', 7, Date.now() / 1000 + 3600);
    const origin = { Origin: 'https://posv3.radianceph.com' };

    assert.equal((await fetch(`${base}/stream?t=bad`, { headers: origin })).status, 401);
    assert.equal((await fetch(`${base}/stream?t=${good}`, { headers: { Origin: 'https://evil.example' } })).status, 403);
    assert.equal((await fetch(`${base}/stream?t=${ticket('nosuchshop', 7, Date.now() / 1000 + 60)}`, { headers: origin })).status, 404);

    const ctl = new AbortController();
    const res = await fetch(`${base}/stream?t=${good}&after=1`, { headers: origin, signal: ctl.signal });
    assert.equal(res.status, 200);
    assert.equal(res.headers.get('content-type'), 'text/event-stream; charset=utf-8');
    assert.equal(res.headers.get('access-control-allow-origin'), 'https://posv3.radianceph.com');
    const reader = res.body.getReader();
    let text = '';
    const until = async (needle) => {
        const end = Date.now() + 5000;
        while (!text.includes(needle) && Date.now() < end) {
            const { value, done } = await reader.read();
            if (done) { break; }
            text += Buffer.from(value).toString('utf8');
        }
    };
    await until('id: 3');
    assert.ok(text.startsWith('retry: 3000'), text);
    assert.ok(!text.includes('id: 1\n'), 'nothing at or before the id the screen has');
    assert.ok(!text.includes('not for 7'), 'only the person\'s own');
    assert.ok(text.includes('id: 3\nevent: chat\ndata: {"thread_id":3}'));
    add.run(7, 'badge', '{"badge":{"notice":2,"chat":0}}');
    await until('id: 4');
    assert.ok(text.includes('id: 4\nevent: badge\ndata: {"badge":{"notice":2,"chat":0}}'), 'a new one within the next round');
    const health = await (await fetch(`${base}/health`)).json();
    assert.equal(health.clients, 1);
    assert.equal(health.shops, 1);
    ctl.abort();
    await new Promise((r) => setTimeout(r, 200));
    assert.equal((await (await fetch(`${base}/health`)).json()).clients, 0, 'a closed screen is let go');
    server.close();
    db.close();
    rmSync(dir, { recursive: true, force: true });
});
