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
 * <meta name="rpos-live" content='{"url":…,"after":<the page's newest event id>,"key":"<shop>:<person>"}'>
 */
(function () {
    'use strict';
    var meta = document.querySelector('meta[name="rpos-live"]');
    if (!meta || !window.EventSource) { return; }
    var cfg;
    try { cfg = JSON.parse(meta.getAttribute('content') || ''); } catch (e) { return; }
    if (!cfg || !cfg.url || !cfg.key) { return; }

    var TYPES = ['notice', 'chat', 'chat_read'];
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

    var open = function () {
        if (source || stopped) { return; }
        source = new EventSource(cfg.url + (cfg.url.indexOf('?') < 0 ? '?' : '&') + 'after=' + last);
        TYPES.forEach(function (type) { source.addEventListener(type, onEvent); });
        source.addEventListener('error', function () {
            // CLOSED: the server said stop (204: off or signed out) or did not answer as a stream; it stays off
            if (source && source.readyState === 2) {
                source = null;
                stopped = true;
                stepDown();
            }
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
