// node --test tools/live-ws.test.mjs   (run on ribs02 after tools/build-js.sh, which installs esbuild)
// ts/rpos-live.ts's line choice (radiance-flow#8), in a bare vm with a fake page, fake EventSource and a fake of the
// vendored client (public/js/lib/flow-live.js, radiance-flow clients/js): the default stays SSE and never loads the
// library; LIVE_TRANSPORT=ws connects to Flow's /ws with topic pos.live, the ticket from live/ticket and the last offset,
// passes the events on as "rpos:live"; two failed connects in a row leave it for the SSE line from the last offset.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import vm from 'node:vm';
import { readFileSync } from 'node:fs';
import { transform } from 'esbuild';

const source = readFileSync(new URL('../ts/rpos-live.ts', import.meta.url), 'utf8');
const { code } = await transform(source, { loader: 'ts', target: 'chrome99' });
const tick = () => new Promise((r) => setImmediate(r));

/** a page with the rpos-live meta; $libOk false makes the library's script fail to load */
function page(cfg, { libOk = true } = {}) {
    const out = { sources: [], lines: [], events: [], timers: [], scripts: [], tickets: 0, fetched: [] };
    class EventSource {
        constructor(url) { this.url = url; this.readyState = 1; out.sources.push(this); }
        addEventListener() {}
        close() { this.readyState = 2; }
    }
    const lib = {
        connect(o) {
            const line = { o, stopped: false, stop() { this.stopped = true; }, offset: o.after };
            out.lines.push(line);
            // the client asks for a ticket at every connect (the first one right here)
            line.ask = () => o.ticket().then((t) => { line.last = t; return t; }, (e) => { line.error = e; });
            line.ask();
            return line;
        },
    };
    const handlers = {};
    const window = {
        EventSource, WebSocket: function WebSocket() {},
        addEventListener() {},
        navigator: {},
    };
    const document = {
        hidden: false,
        head: { appendChild(tag) {
            out.scripts.push(tag.src);
            setImmediate(() => { if (libOk) { window.RadianceFlowLive = lib; tag.onload(); } else { tag.onerror(); } });
        } },
        createElement: () => ({}),
        querySelector: () => ({ getAttribute: () => JSON.stringify(cfg) }),
        querySelectorAll: () => [],
        addEventListener(name, fn) { handlers[name] = fn; },
        dispatchEvent(ev) { out.events.push([ev.type, ev.detail]); },
    };
    const context = {
        window, document, navigator: window.navigator, EventSource, WebSocket: window.WebSocket, console,
        CustomEvent: class { constructor(type, init) { this.type = type; this.detail = init.detail; } },
        BroadcastChannel: undefined, AbortController,
        fetch: (url) => { out.fetched.push(url); out.tickets++; return Promise.resolve({ status: 200, json: () => Promise.resolve({ t: 'TICKET-' + out.tickets, ws: cfg.ws }) }); },
        setTimeout: (fn, ms) => { if (ms === 0) { setImmediate(fn); } else { out.timers.push([fn, ms]); } return out.timers.length; },
        clearTimeout: () => {}, parseInt, Promise, JSON,
    };
    window.document = document;
    window.fetch = context.fetch;
    out.window = window;
    vm.runInNewContext(code, context);

    return out;
}

const base = { url: '/live', after: 40, key: 'demo:7' };
const ws = { ...base, transport: 'ws', ws: 'wss://live.example.test/ws', ticket: '/live/ticket', lib: '/js/lib/flow-live.js' };

test('the default is the SSE line and the library is never loaded', async () => {
    const p = page({ ...base, ticket: '/live/ticket' });
    await tick();
    assert.equal(p.sources.length, 1);
    assert.equal(p.sources[0].url, '/live?after=40');
    assert.deepEqual(p.scripts, []);
    assert.equal(p.lines.length, 0);
});

test('ws: connects to /ws with the topic, the last offset and a ticket, and passes the events on', async () => {
    const p = page(ws);
    await tick(); await tick();
    assert.deepEqual(p.scripts, ['/js/lib/flow-live.js']);
    assert.equal(p.sources.length, 0, 'no SSE line while the socket is used');
    const [line] = p.lines;
    assert.equal(line.o.url, 'wss://live.example.test/ws');
    assert.equal(line.o.topic, 'pos.live');
    assert.equal(line.o.after, 40);
    assert.deepEqual(p.fetched, ['/live/ticket']);
    assert.equal(line.last, 'TICKET-1');
    line.o.onState('ws');
    line.o.onEvent({ id: 41, type: 'notice', data: { notice_id: 3 }, at: 1 });
    line.o.onEvent({ id: 42, type: 'unknown_type', data: {}, at: 1 });
    line.o.onEvent({ id: 43, type: 'chat', data: { thread_id: 2 }, at: 1 });
    assert.deepEqual(p.events.map(([t, d]) => [t, d.id]), [['rpos:live', 41], ['rpos:live:notice', 41], ['rpos:live', 43], ['rpos:live:chat', 43]]);
    assert.equal(p.window.rposLive.last(), 43, 'the resume point follows the events');
});

test('ws: two failed connects in a row leave the socket for the SSE line, from the last offset', async () => {
    const p = page(ws);
    await tick(); await tick();
    const [line] = p.lines;
    line.o.onEvent({ id: 50, type: 'badge', data: {}, at: 1 });
    await line.ask(); // the second connect: allowed (one failure so far)
    assert.equal(p.sources.length, 0);
    await line.ask(); // the third: two in a row failed
    await tick(); await tick();
    assert.ok(line.error, 'its ticket was refused');
    assert.equal(line.stopped, true, 'the socket is let go');
    assert.equal(p.sources.length, 1);
    assert.equal(p.sources[0].url, '/live?after=50');
    assert.ok(p.timers.some(([, ms]) => ms === 300000), 'the socket again in 5 minutes');
});

test('ws: a socket that held resets the count', async () => {
    const p = page(ws);
    await tick(); await tick();
    const [line] = p.lines;
    await line.ask();
    line.o.onState('ws'); // subscribed: it held
    await line.ask();
    await line.ask();
    await tick();
    assert.equal(p.sources.length, 0, 'two since it held is the limit; not yet');
    assert.equal(line.stopped, false);
});

test('ws: a library that does not load goes straight to the SSE line', async () => {
    const p = page(ws, { libOk: false });
    await tick(); await tick();
    assert.equal(p.lines.length, 0);
    assert.equal(p.sources.length, 1);
    assert.equal(p.sources[0].url, '/live?after=40');
});
