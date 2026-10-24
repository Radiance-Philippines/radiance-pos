// node --test live-hub/test-push.mjs: the hub as it runs on the VPS (LIVE_SOURCE=push). A push is taken only with a
// good signature (the same bytes tools/live-forward.php signs) and a fresh time; its events go to the person's open
// screens at once, and a screen that comes back gets the ones it missed from the buffer, nothing of anyone else's.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createHmac } from 'node:crypto';

const SECRET = 'k'.repeat(40);
process.env.LIVE_SECRET = SECRET;
process.env.LIVE_SOURCE = 'push';
process.env.ALLOWED_ORIGINS = 'https://posv3.radianceph.com';
process.env.LIVE_NO_LISTEN = '1';
const { verifyPush, server } = await import('./server.mjs');

const b64 = (s) => Buffer.from(s).toString('base64').replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
const ticket = (shop, person) => {
    const body = b64(JSON.stringify({ s: shop, p: person, e: Date.now() / 1000 + 3600 }));
    return body + '.' + b64(createHmac('sha256', SECRET).update(body).digest());
};
const sign = (body, time = Math.floor(Date.now() / 1000)) => ({ 'X-Live-Time': String(time), 'X-Live-Signature': createHmac('sha256', SECRET).update(`${time}.${body}`).digest('hex') });

test('a push signed by tools/live-forward.php is taken', () => {
    // rpos_forward_sign('{"shops":{}}', str_repeat('k', 40), 1700000000)
    assert.equal(verifyPush('1700000000', '20dc90a2e9e5a5a23054bac725ad6397cdf79d058b79689c64b74e9665148483', '{"shops":{}}', SECRET, 1700000000), true);
    assert.equal(verifyPush('1700000000', '20dc90a2e9e5a5a23054bac725ad6397cdf79d058b79689c64b74e9665148483', '{"shops":{}}', SECRET, 1700000500), false, 'too old');
    assert.equal(verifyPush('1700000000', '20dc90a2e9e5a5a23054bac725ad6397cdf79d058b79689c64b74e9665148483', '{"shops":{"x":[]}}', SECRET, 1700000000), false, 'another body');
});

test('pushed events reach the person\'s screen, and a returning screen catches up', async () => {
    await new Promise((r) => server.listen(0, r));
    const base = `http://127.0.0.1:${server.address().port}`;
    const origin = { Origin: 'https://posv3.radianceph.com' };
    const post = (shops, headers) => {
        const body = JSON.stringify({ shops });
        return fetch(`${base}/push`, { method: 'POST', body, headers: { 'Content-Type': 'application/json', ...(headers || sign(body)) } });
    };
    assert.equal((await post({ demo: [] }, { 'X-Live-Time': '1', 'X-Live-Signature': 'x' })).status, 401, 'unsigned');
    assert.equal((await post({ demo: [{ id: 1, person: 7, type: 'notice', payload: { notice_id: 1 } }] })).status, 200);

    const ctl = new AbortController();
    const res = await fetch(`${base}/stream?t=${ticket('demo', 7)}&after=1`, { headers: origin, signal: ctl.signal });
    assert.equal(res.status, 200);
    const reader = res.body.getReader();
    let text = '';
    const until = async (needle) => {
        const end = Date.now() + 4000;
        while (!text.includes(needle) && Date.now() < end) {
            const { value, done } = await reader.read();
            if (done) { break; }
            text += Buffer.from(value).toString('utf8');
        }
    };
    const r2 = await post({ demo: [{ id: 2, person: 8, type: 'chat', payload: { secret: 'not for 7' } }, { id: 3, person: 7, type: 'chat', payload: { thread_id: 4 } }] });
    assert.deepEqual(await r2.json(), { ok: true, taken: 2 });
    await until('id: 3');
    assert.ok(text.includes('id: 3\nevent: chat\ndata: {"thread_id":4}'), text);
    assert.ok(!text.includes('not for 7'));
    assert.ok(!text.includes('id: 1\n'), 'nothing at or before the screen\'s id');
    ctl.abort();
    // gone for a moment; meanwhile one more for 7; the screen comes back from id 3
    await post({ demo: [{ id: 5, person: 7, type: 'badge', payload: { badge: { notice: 1, chat: 0 } } }] });
    const again = await fetch(`${base}/stream?t=${ticket('demo', 7)}&after=3`, { headers: origin });
    const r = again.body.getReader();
    let back = '';
    const end = Date.now() + 3000;
    while (!back.includes('id: 5') && Date.now() < end) {
        const { value, done } = await r.read();
        if (done) { break; }
        back += Buffer.from(value).toString('utf8');
    }
    assert.ok(back.includes('id: 5\nevent: badge'), 'caught up from the buffer');
    assert.equal((await post({ demo: [{ id: 4, person: 7, type: 'chat', payload: {} }] }).then((x) => x.json())).taken, 0, 'an older id is not taken twice');
    const health = await (await fetch(`${base}/health`)).json();
    assert.equal(health.source, 'push');
    // /status (admin.radianceph.com, through tools/live-forward.php): signed, counts only, no event content
    assert.equal((await fetch(`${base}/status`)).status, 401, 'unsigned');
    const st = await (await fetch(`${base}/status`, { headers: sign('status') })).json();
    assert.equal(st.ok, true);
    assert.equal(st.lines, 1);
    assert.deepEqual([st.shops.demo.lines, st.shops.demo.people, st.shops.demo.lastEvent], [1, 1, 5]);
    assert.equal(st.counts.pushes, 4);
    assert.equal(st.counts.badPushes, 1);
    assert.equal(st.caps.perPerson, 8);
    assert.ok(st.memory.rss > 0 && st.machine.cpus > 0 && st.loop && 'p99' in st.loop);
    assert.ok(!JSON.stringify(st).includes('thread_id') && !JSON.stringify(st).includes('not for 7'), 'no event content');
    assert.equal((await fetch(`${base}/status`, { headers: sign('status', Math.floor(Date.now() / 1000) - 600) })).status, 401, 'too old');
    server.closeAllConnections();
    server.close();
});
