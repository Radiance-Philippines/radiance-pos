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
 * - With the live hub on for the shop (cfg.hub: radiance-hub, one Node.js process for every shop's lines), the
 *   line is held there; a ticket that ran out is renewed from cfg.ticket; a hub that does not answer three times in a
 *   row is left for posv3's own line (cfg.url).
 * - The hub is radiance-hub (https://hub.radianceph.com, app "pos"); it replaced Radiance Flow's WebSocket line (LIVE_TRANSPORT=ws,
 *   removed 2026-12-07). A hub that is down is never a blocker: after three misses the screen holds posv3's own line
 *   (cfg.url) and tries the hub again in 5 minutes; with neither, the screens keep to their own refresh.
 * <meta name="rpos-live" content='{"url":…,"after":<the page's newest event id>,"key":"<shop>:<person>", "hub"?, "ticket"?}'>
 */
(function () {
    'use strict';
    // what this file reads of the rpos-live meta (modules/templates/Templates.php): after, the newest event id (a number
    // the code reads with parseInt); hub and ticket only with the live hub on
    interface LiveConfig { url: string; after: number | string; key: string; hub?: string; ticket?: string }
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

    // the live hub (radiance-hub): one process for every shop's lines, no PHP worker; posv3's own line
    // (cfg.url) when the shop does not use it or it cannot be reached
    var hubMisses = 0;
    var useHub = !!cfg.hub;
    var open = function () {
        if (source || stopped) { return; }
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
