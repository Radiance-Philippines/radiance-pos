/*
 * Live updates in the browser (#30): one stream per browser for this shop and person, not one per tab.
 * - The tab holding the Web Lock opens the stream (GET live, modules/live) and passes every event to the shop's
 *   other tabs over a BroadcastChannel. When it closes, or is hidden for a minute, it lets go and a visible tab
 *   takes over from the last event id seen, so nothing is missed. With every tab hidden there is no stream; the
 *   first one shown again catches up (the events wait on the server for 7 days).
 * - A browser without Web Locks streams from each visible tab (the same rules otherwise).
 * - EventSource reconnects by itself after each 25 s stream (Last-Event-ID), and polls every 15 s when the
 *   account's stream slots are full (the server says so); a 204 (live updates off, signed out) stops it for good.
 * - Each event is dispatched on document as "rpos:live" and "rpos:live:<type>" ({id, type, data}); the Notice badge,
 *   the board and the chat listen there. The badges' numbers come from the server with each event.
 * - With the live hub on for the shop (cfg.hub: live-hub/server.mjs, one Node.js process for every shop's lines), the
 *   line is held there; a ticket that ran out is renewed from cfg.ticket; a hub that does not answer three times in a
 *   row is left for posv3's own line (cfg.url).
 * - With LIVE_TRANSPORT=ws for the shop (cfg.transport "ws", radiance-flow#8) the line is a WebSocket to Radiance Flow's /ws
 *   (cfg.ws), through the vendored protobuf-es client (lib/flow-live.js, loaded from cfg.lib only then): it subscribes to
 *   topic pos.live with the Live_hub ticket from cfg.ticket (GET live/ticket: {"t", "ws"}), resumes from the last event id
 *   seen, and reconnects with backoff. A socket that cannot be held twice in a row (or a library that does not load) goes
 *   to the SSE line above, and the socket is tried again in 5 minutes. Same events, same callbacks, same tab sharing.
 * <meta name="rpos-live" content='{"url":…,"after":<the page's newest event id>,"key":"<shop>:<person>", "hub"?, "ticket"?,
 *   "transport"?:"ws", "ws"?, "lib"?}'>
 */
(function () {
    'use strict';
    // what this file reads of the rpos-live meta (modules/templates/Templates.php): after, the newest event id (a number
    // the code reads with parseInt); hub and ticket only with the live hub on
    interface LiveConfig { url: string; after: number | string; key: string; hub?: string; ticket?: string; transport?: string; ws?: string; lib?: string }
    // what this file uses of the vendored client (public/js/lib/flow-live.js, radiance-flow clients/js: LiveLine/connect)
    interface FlowLiveMessage { id: number; type: string; data: unknown; at: number }
    interface FlowLiveLine { stop: () => void; readonly offset: number }
    interface FlowLiveLib {
        connect: (o: { url: string; ticket: () => Promise<string>; topic?: string; after?: number; onEvent: (m: FlowLiveMessage) => void; onState?: (s: 'ws' | 'poll' | 'down') => void }) => FlowLiveLine;
    }
    var meta = document.querySelector('meta[name="rpos-live"]');
    if (!meta || !window.EventSource) { return; }
    var cfg: LiveConfig;
    try { cfg = JSON.parse(meta.getAttribute('content') || ''); } catch (e) { return; }
    if (!cfg || !cfg.url || !cfg.key) { return; }

    // the types the server sends (Events::emit / emit_with_badges; tests/LiveTypesTest): an EventSource drops a named
    // event nobody listens to. "badge": a read on another tab or device (Chat.php, Home.php), its counts in the payload
    var TYPES: RposLiveType[] = ['notice', 'chat', 'badge', 'scan'];
    var HIDDEN_GRACE_MS = 60000;
    var name = 'rpos-live:' + cfg.key;
    var last = parseInt(cfg.after as string, 10) || 0;
    var delivered: Record<number, boolean> = {};
    var channel = window.BroadcastChannel ? new BroadcastChannel(name) : null;
    var source: EventSource | null = null;
    var release: (() => void) | null = null;
    var waiting: AbortController | null = null;
    var hiddenTimer: number | null = null;
    var stopped = false;

    var deliver = function (ev: RposLiveEvent) {
        if (!ev || !ev.id || delivered[ev.id]) { return; }
        delivered[ev.id] = true;
        if (ev.id > last) { last = ev.id; }
        document.dispatchEvent(new CustomEvent('rpos:live', { detail: ev }));
        document.dispatchEvent(new CustomEvent('rpos:live:' + ev.type, { detail: ev }));
    };

    var onEvent = function (e: MessageEvent<string>) {
        var data: unknown = {};
        try { data = JSON.parse(e.data || '{}'); } catch (err) { return; }
        var ev: RposLiveEvent = { id: parseInt(e.lastEventId, 10) || 0, type: e.type as RposLiveType, data: data };
        deliver(ev);
        if (channel) { channel.postMessage(ev); }
    };

    // the live hub (live-hub/server.mjs): one process for every shop's lines, no PHP worker; posv3's own line
    // (cfg.url) when the shop does not use it or it cannot be reached
    var hubMisses = 0;
    var useHub = !!cfg.hub;
    var open = function () {
        if (source || line || wsOpening || stopped) { return; }
        if (useWs) { openWs(); return; }
        var hub = useHub && cfg.hub;
        var base = hub ? cfg.hub! : cfg.url;
        var opened = false;
        source = new EventSource(base + (base.indexOf('?') < 0 ? '?' : '&') + 'after=' + last);
        TYPES.forEach(function (type) { source!.addEventListener(type, onEvent); });
        source.addEventListener('open', function () { opened = true; hubMisses = 0; });
        source.addEventListener('error', function () {
            if (!source) { return; }
            // a line that was open and dropped counts from its next try; tries that never open add up
            var missed = hub && !opened;
            opened = false;
            if (missed && ++hubMisses >= 3) {
                // the hub does not answer: posv3's own line, and the hub again in 5 minutes
                close();
                useHub = false;
                hubMisses = 0;
                open();
                setTimeout(function () {
                    if (stopped || useHub || !cfg.hub) { return; }
                    useHub = true;
                    if (source) { close(); open(); }
                }, 300000);
                return;
            }
            if (source.readyState !== 2) { return; }
            source = null;
            if (hub && cfg.ticket) {
                // the hub said no (its ticket ran out, 401): a new ticket from posv3, else posv3's own line
                fetch(cfg.ticket, { credentials: 'same-origin', headers: { 'HX-Request': 'true' } })
                    .then(function (r) { return r.status === 200 ? r.json() : null; })
                    .then(function (json: { hub?: string } | null) {
                        if (json && json.hub) { cfg.hub = json.hub; } else { useHub = false; }
                        open();
                    })
                    .catch(function () { useHub = false; open(); });
                return;
            }
            // CLOSED: the server said stop (204: off or signed out) or did not answer as a stream; it stays off
            stopped = true;
            stepDown();
        });
    };

    var close = function () {
        if (source) { source.close(); source = null; }
        closeWs();
    };

    // the WebSocket line to Radiance Flow (LIVE_TRANSPORT=ws): the vendored client holds the socket, resumes by offset and
    // reconnects with backoff; this only decides when it has failed enough to leave it for the SSE line
    var useWs = cfg.transport === 'ws' && !!cfg.ws && !!cfg.ticket && !!window.WebSocket;
    var line: FlowLiveLine | null = null;
    var wsOpening = false;
    var wsGen = 0;
    var libWaiting: ((lib: FlowLiveLib | null) => void)[] | null = null;

    var withLib = function (done: (lib: FlowLiveLib | null) => void) {
        var have = (window as unknown as { RadianceFlowLive?: FlowLiveLib }).RadianceFlowLive;
        if (have) { done(have); return; }
        if (libWaiting) { libWaiting.push(done); return; }
        libWaiting = [done];
        var finish = function () {
            var waiting = libWaiting || [];
            libWaiting = null;
            var lib = (window as unknown as { RadianceFlowLive?: FlowLiveLib }).RadianceFlowLive || null;
            waiting.forEach(function (fn) { fn(lib); });
        };
        var tag = document.createElement('script');
        tag.src = cfg.lib || '';
        tag.onload = finish;
        tag.onerror = finish;
        document.head.appendChild(tag);
    };

    var fetchTicket = function (): Promise<string> {
        return fetch(cfg.ticket!, { credentials: 'same-origin', headers: { 'HX-Request': 'true' } })
            .then(function (r) { return r.status === 200 ? r.json() : Promise.reject(new Error('ticket ' + r.status)); })
            .then(function (json: { t?: string }) { return json && json.t ? json.t : Promise.reject(new Error('no ticket')); });
    };

    var closeWs = function () {
        wsGen++;
        wsOpening = false;
        if (line) { line.stop(); line = null; }
    };

    // the socket could not be held: the SSE line (what the shop had before), and the socket again in 5 minutes
    var wsDown = function () {
        closeWs();
        useWs = false;
        if (!stopped) { open(); }
        setTimeout(function () {
            if (stopped || useWs) { return; }
            useWs = true;
            if (source) { close(); open(); }
        }, 300000);
    };

    var openWs = function () {
        if (line || wsOpening || stopped) { return; }
        wsOpening = true;
        var mine = ++wsGen;
        withLib(function (lib) {
            wsOpening = false;
            if (mine !== wsGen || stopped) { return; } // let go (hidden, left) while the library loaded
            if (!lib) { wsDown(); return; }
            // connects tried since the socket last held: the third one means two in a row failed
            var tries = 0;
            line = lib.connect({
                url: cfg.ws!,
                topic: 'pos.live',
                after: last,
                ticket: function () {
                    if (tries++ >= 2) {
                        setTimeout(wsDown, 0);
                        return Promise.reject(new Error('socket down'));
                    }
                    return fetchTicket();
                },
                onState: function (state) { if (state === 'ws') { tries = 0; } },
                onEvent: function (m) {
                    if (TYPES.indexOf(m.type as RposLiveType) < 0) { return; }
                    var ev: RposLiveEvent = { id: m.id, type: m.type as RposLiveType, data: m.data };
                    deliver(ev);
                    if (channel) { channel.postMessage(ev); }
                }
            });
        });
    };

    var stepDown = function () {
        close();
        if (waiting) { waiting.abort(); waiting = null; }
        if (release) { release(); release = null; }
    };

    var lead = function () {
        if (stopped || document.hidden) { return; }
        if (!navigator.locks || !window.AbortController) { open(); return; }
        if (release || waiting) { return; }
        waiting = new AbortController();
        navigator.locks.request(name, { signal: waiting.signal }, function () {
            waiting = null;
            return new Promise<void>(function (resolve) {
                release = resolve;
                open();
            });
        }).catch(function () { /* aborted: this tab was hidden or left before its turn */ });
    };

    if (channel) {
        channel.onmessage = function (e: MessageEvent<RposLiveEvent>) { deliver(e.data); };
    }

    document.addEventListener('visibilitychange', function () {
        if (document.hidden) {
            clearTimeout(hiddenTimer!); // (null too: nothing to clear)
            hiddenTimer = setTimeout(stepDown, HIDDEN_GRACE_MS);
        } else {
            clearTimeout(hiddenTimer!);
            lead();
        }
    });
    window.addEventListener('pagehide', stepDown);
    window.addEventListener('pageshow', function (e) { if (e.persisted) { lead(); } });

    // the shared helpers the badges and the chat use
    window.rposLive = {
        last: function () { return last; },
        badge: function (selector, count) {
            document.querySelectorAll<HTMLElement>(selector).forEach(function (el) {
                var n = Math.max(0, parseInt(count as string, 10) || 0); // (a number too: parseInt reads its String())
                el.textContent = n > 99 ? '99+' : String(n);
                el.hidden = n === 0;
                if (n > 0) {
                    el.classList.remove('rpos-badge-pop');
                    void el.offsetWidth;
                    el.classList.add('rpos-badge-pop');
                }
            });
        }
    };

    lead();
})();
