// radiance-pos live hub (owner, 2026-10-24: "does event loop helps here????", "a dedicated cron that switches each
// shop to process" -> "Build it, trial on demo first"). One always-on Node.js process (an event loop) holds every
// screen's live line for every shop, so the lines cost no PHP worker on the shops' website (posv3). Once a second it
// goes shop by shop: the shops with screens open are read (their pos.sqlite, read-only, WAL: never in a cashier's
// way) for the new rows of rpos_events (core/Events.php) of the people watching, and each row goes to that person's
// screens as a server-sent event, exactly as modules/live does it in PHP.
//
//   GET /stream?t=<ticket>&after=<event id>   the live line; the ticket comes from posv3 (modules/live: live/ticket)
//   GET /health                               {ok, clients, shops, up}
//
// A ticket is <base64url JSON {s: shop, p: person, e: expiry (unix s)}>.<base64url HMAC-SHA256 of the first part>,
// signed with the secret posv3 shares (LIVE_SECRET, or "secret" in LIVE_CONFIG). A screen gets its own person's
// events of its own shop, nothing else. No dependencies: node:http, node:crypto, node:sqlite (Node 22.13+ / 24).
import http from 'node:http';
import { createHmac, timingSafeEqual } from 'node:crypto';
import { DatabaseSync } from 'node:sqlite';
import { existsSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import { homedir } from 'node:os';

const env = process.env;
const fileConfig = (() => {
    const path = env.LIVE_CONFIG || join(homedir(), 'radiance-pos', 'run', 'live-hub.json');
    try { return JSON.parse(readFileSync(path, 'utf8')); } catch { return {}; }
})();
const SECRET = env.LIVE_SECRET || fileConfig.secret || '';
const TENANTS = env.TENANTS_DIR || fileConfig.tenants || join(homedir(), 'radiance-pos', 'tenants');
const ORIGINS = (env.ALLOWED_ORIGINS || fileConfig.origins || 'https://posv3.radianceph.com').split(',').map((o) => o.trim()).filter(Boolean);
const PORT = Number(env.PORT || 3000);
const TICK_MS = 1000;
const HEARTBEAT_MS = 15000;
const IDLE_CLOSE_MS = 60000;
const MAX_CLIENTS = Number(env.LIVE_MAX_CLIENTS || 3000);
const MAX_PER_PERSON = 8;
const BATCH = 500;

if (SECRET.length < 32) {
    console.error('live-hub: no secret (LIVE_SECRET or live-hub.json "secret", 32+ characters)');
    process.exit(1);
}

/** shop slug -> {db, stmt, clients: Set, idleSince} */
const shops = new Map();
let clientCount = 0;
const started = Date.now();

const b64url = (buf) => Buffer.from(buf).toString('base64').replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');

/** The ticket's {shop, person} when its signature and expiry hold, else null */
export function verifyTicket(ticket, secret = SECRET, now = Date.now() / 1000) {
    if (typeof ticket !== 'string' || ticket.length > 512 || !ticket.includes('.')) { return null; }
    const [body, sig] = ticket.split('.', 2);
    const want = b64url(createHmac('sha256', secret).update(body).digest());
    const a = Buffer.from(sig || '');
    const b = Buffer.from(want);
    if (a.length !== b.length || !timingSafeEqual(a, b)) { return null; }
    let data;
    try { data = JSON.parse(Buffer.from(body.replace(/-/g, '+').replace(/_/g, '/'), 'base64').toString('utf8')); } catch { return null; }
    if (!data || typeof data.s !== 'string' || !/^[a-z0-9_-]{1,64}$/.test(data.s) || !Number.isInteger(data.p) || data.p <= 0 || !Number.isFinite(data.e) || data.e < now) { return null; }
    return { shop: data.s, person: data.p };
}

function shopFor(slug) {
    let shop = shops.get(slug);
    if (shop) { return shop; }
    const file = join(TENANTS, slug, 'pos.sqlite');
    if (!existsSync(file)) { return null; }
    const db = new DatabaseSync(file, { readOnly: true });
    shop = {
        db,
        // the rows after an id for the people watching (a JSON list), oldest first
        after: db.prepare('SELECT event_id, person_id, type, payload FROM rpos_events WHERE event_id > ? AND person_id IN (SELECT value FROM json_each(?)) ORDER BY event_id LIMIT ' + BATCH),
        latest: db.prepare('SELECT COALESCE(MAX(event_id), 0) AS id FROM rpos_events WHERE person_id = ?'),
        clients: new Set(),
        idleSince: 0,
    };
    shops.set(slug, shop);
    return shop;
}

function closeShop(slug, shop) {
    try { shop.db.close(); } catch { /* already closed */ }
    shops.delete(slug);
}

function frame(row) {
    const type = String(row.type).replace(/[^a-z_]/g, '');
    let data = '{}';
    try { data = JSON.stringify(JSON.parse(row.payload)); } catch { /* a broken row goes as {} */ }
    return `id: ${row.event_id}\nevent: ${type}\ndata: ${data}\n\n`;
}

// shop by shop, once a second: what is new for the people watching
setInterval(() => {
    const now = Date.now();
    for (const [slug, shop] of shops) {
        if (shop.clients.size === 0) {
            if (!shop.idleSince) { shop.idleSince = now; }
            if (now - shop.idleSince > IDLE_CLOSE_MS) { closeShop(slug, shop); }
            continue;
        }
        shop.idleSince = 0;
        let from = Infinity;
        const people = new Set();
        for (const c of shop.clients) { from = Math.min(from, c.last); people.add(c.person); }
        let rows;
        try {
            rows = shop.after.all(from, JSON.stringify([...people]));
        } catch (e) {
            console.error(`live-hub ${slug}: ${e.message}`);
            for (const c of shop.clients) { c.res.end(); }
            closeShop(slug, shop);
            continue;
        }
        for (const row of rows) {
            for (const c of shop.clients) {
                if (c.person === row.person_id && row.event_id > c.last) {
                    c.res.write(frame(row));
                    c.last = row.event_id;
                    c.wrote = now;
                }
            }
        }
    }
}, TICK_MS).unref();

// a comment line now and then, so no proxy sees an idle line
setInterval(() => {
    const now = Date.now();
    for (const shop of shops.values()) {
        for (const c of shop.clients) {
            if (now - c.wrote >= HEARTBEAT_MS) { c.res.write(': hb\n\n'); c.wrote = now; }
        }
    }
}, 5000).unref();

function cors(req, res) {
    const origin = req.headers.origin;
    if (origin && ORIGINS.includes(origin)) {
        res.setHeader('Access-Control-Allow-Origin', origin);
        res.setHeader('Vary', 'Origin');
        return true;
    }
    return !origin;
}

const server = http.createServer((req, res) => {
    const url = new URL(req.url, 'http://hub');
    res.setHeader('X-Content-Type-Options', 'nosniff');
    if (url.pathname === '/health') {
        res.writeHead(200, { 'Content-Type': 'application/json', 'Cache-Control': 'no-store' });
        res.end(JSON.stringify({ ok: true, clients: clientCount, shops: shops.size, up: Math.round((Date.now() - started) / 1000) }));
        return;
    }
    if (url.pathname !== '/stream' || req.method !== 'GET') {
        res.writeHead(404).end();
        return;
    }
    if (!cors(req, res)) {
        res.writeHead(403).end();
        return;
    }
    const who = verifyTicket(url.searchParams.get('t'));
    if (!who) {
        // the screen asks posv3 for a new ticket (rpos-live.js)
        res.writeHead(401, { 'Cache-Control': 'no-store' }).end();
        return;
    }
    if (clientCount >= MAX_CLIENTS) {
        res.writeHead(503, { 'Retry-After': '15' }).end();
        return;
    }
    let shop;
    try { shop = shopFor(who.shop); } catch (e) { console.error(`live-hub ${who.shop}: ${e.message}`); shop = null; }
    if (!shop) {
        res.writeHead(404).end();
        return;
    }
    let mine = 0;
    for (const c of shop.clients) { if (c.person === who.person) { mine++; } }
    if (mine >= MAX_PER_PERSON) {
        res.writeHead(429, { 'Retry-After': '15' }).end();
        return;
    }
    let last = Math.max(Number(req.headers['last-event-id']) || 0, Number(url.searchParams.get('after')) || 0);
    if (last <= 0) {
        try { last = Number(shop.latest.get(who.person).id) || 0; } catch { last = 0; }
    }
    res.writeHead(200, {
        'Content-Type': 'text/event-stream; charset=utf-8',
        'Cache-Control': 'no-cache, no-store, no-transform',
        'X-Accel-Buffering': 'no',
        Connection: 'keep-alive',
    });
    res.write('retry: 3000\n\n');
    const client = { res, person: who.person, last, wrote: Date.now() };
    shop.clients.add(client);
    clientCount++;
    req.socket.setTimeout(0);
    req.socket.setKeepAlive(true, 30000);
    const gone = () => {
        if (shop.clients.delete(client)) { clientCount--; }
    };
    req.on('close', gone);
    res.on('error', gone);
});

server.keepAliveTimeout = 0;
server.requestTimeout = 0;
server.headersTimeout = 15000;
if (env.LIVE_NO_LISTEN !== '1') {
    server.listen(PORT, () => console.log(`live-hub on :${PORT}, tenants ${TENANTS}, origins ${ORIGINS.join(' ')}`));
}
export { server };
