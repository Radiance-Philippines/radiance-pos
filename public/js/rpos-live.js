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
 * <meta name="rpos-live" content='{"url":…,"after":<the page's newest event id>,"key":"<shop>:<person>", "hub"?, "ticket"?}'>
 */
(function () {
    'use strict';
    var meta = document.querySelector('meta[name="rpos-live"]');
    if (!meta || !window.EventSource) { return; }
    var cfg;
    try { cfg = JSON.parse(meta.getAttribute('content') || ''); } catch (e) { return; }
    if (!cfg || !cfg.url || !cfg.key) { return; }

    var TYPES = ['notice', 'chat', 'chat_read', 'scan'];
    var HIDDEN_GRACE_MS = 60000;
    var name = 'rpos-live:' + cfg.key;
    var last = parseInt(cfg.after, 10) || 0;
    var delivered = {};
    var channel = window.BroadcastChannel ? new BroadcastChannel(name) : null;
    var source = null;
    var release = null;
    var waiting = null;
    var hiddenTimer = null;
    var stopped = false;

    var deliver = function (ev) {
        if (!ev || !ev.id || delivered[ev.id]) { return; }
        delivered[ev.id] = true;
        if (ev.id > last) { last = ev.id; }
        document.dispatchEvent(new CustomEvent('rpos:live', { detail: ev }));
        document.dispatchEvent(new CustomEvent('rpos:live:' + ev.type, { detail: ev }));
    };

    var onEvent = function (e) {
        var data = {};
        try { data = JSON.parse(e.data || '{}'); } catch (err) { return; }
        var ev = { id: parseInt(e.lastEventId, 10) || 0, type: e.type, data: data };
        deliver(ev);
        if (channel) { channel.postMessage(ev); }
    };

    // the live hub (live-hub/server.mjs): one process for every shop's lines, no PHP worker; posv3's own line
    // (cfg.url) when the shop does not use it or it cannot be reached
    var hubMisses = 0;
    var useHub = !!cfg.hub;
    var open = function () {
        if (source || stopped) { return; }
        var hub = useHub && cfg.hub;
        var base = hub ? cfg.hub : cfg.url;
        var opened = false;
        source = new EventSource(base + (base.indexOf('?') < 0 ? '?' : '&') + 'after=' + last);
        TYPES.forEach(function (type) { source.addEventListener(type, onEvent); });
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
                    .then(function (json) {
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
            return new Promise(function (resolve) {
                release = resolve;
                open();
            });
        }).catch(function () { /* aborted: this tab was hidden or left before its turn */ });
    };

    if (channel) {
        channel.onmessage = function (e) { deliver(e.data); };
    }

    document.addEventListener('visibilitychange', function () {
        if (document.hidden) {
            clearTimeout(hiddenTimer);
            hiddenTimer = setTimeout(stepDown, HIDDEN_GRACE_MS);
        } else {
            clearTimeout(hiddenTimer);
            lead();
        }
    });
    window.addEventListener('pagehide', stepDown);
    window.addEventListener('pageshow', function (e) { if (e.persisted) { lead(); } });

    // the shared helpers the badges and the chat use
    window.rposLive = {
        last: function () { return last; },
        badge: function (selector, count) {
            document.querySelectorAll(selector).forEach(function (el) {
                var n = Math.max(0, parseInt(count, 10) || 0);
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
