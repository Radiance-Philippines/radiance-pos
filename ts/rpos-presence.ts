/*
 * Who is online in the staff chat (owner, 2026-10-25: "add online / active presence"; #105).
 * - The heartbeat: while a POS page is in front of the person (the tab visible), the browser tells the shop about once
 *   a minute (POST chat/presence; modules/chat/lib/Chat_presence::touch writes at most once a minute per person). One
 *   beat for all of the person's tabs in this browser (the time of the last one is kept in localStorage); a hidden tab,
 *   a locked phone or a closed laptop sends nothing, so they show "Active 5 min ago" two minutes later. Radiance's
 *   "super" sends none (never shown as online).
 * - While the chat is open, every 30 s the same request asks who the person may see online, and every green dot
 *   ([data-rpos-presence="<id>"] circles), every "Online" / "Active 5 min ago" ([data-rpos-presence-text]) and the
 *   branch's "6 people · 3 online" ([data-rpos-presence-count]) follow, without a reload; then "rpos:presence" (the
 *   map) for the "@" list (rpos-chat.js).
 * Never in a sale's way: a small background request nothing waits on; the server lets the session go at once, and skips
 * the beat when the shop file is busy. Live updates off for the shop (Settings): no presence at all (no config).
 * <meta name="rpos-live" content='{…, "key": "<shop>:<person>", "presence": {"url", "beat", "every", "poll"}}'>
 */
(function () {
    'use strict';
    // what this file reads of the rpos-live meta (modules/templates/Templates.php::presence): every and poll in seconds,
    // numbers the code reads with parseInt
    interface PresenceConfig { key?: string; presence?: { url: string; beat: boolean; every: number | string; poll: number | string } }
    var meta = document.querySelector('meta[name="rpos-live"]');
    var cfg: PresenceConfig | null = null;
    try { cfg = JSON.parse((meta && meta.getAttribute('content')) || 'null'); } catch (e) { cfg = null; }
    var p = cfg && cfg.presence;
    if (!p || !p.url || !window.fetch || !window.FormData) { return; }

    var EVERY = (parseInt(p.every as string, 10) || 65) * 1000;
    var POLL = (parseInt(p.poll as string, 10) || 30) * 1000;
    var KEY = 'rpos-presence:' + (cfg!.key || '');
    var map: RposPresenceMap = {};
    var memo = 0;
    var busy = false;
    var lastPoll = 0;
    var wasOpen = false;
    var stopped = false;

    var stamp = function () {
        // (none kept yet: parseInt(null) is NaN, so 0)
        try { return parseInt(window.localStorage.getItem(KEY)!, 10) || 0; } catch (e) { return memo; }
    };
    var mark = function (t: number) {
        memo = t;
        try { window.localStorage.setItem(KEY, String(t)); } catch (e) { /* private mode: this tab's own time */ }
    };
    var csrf = function () { var m = document.querySelector('meta[name="csrf-token"]'); return m ? m.getAttribute('content')! : ''; };
    var chatOpen = function () { return !!document.querySelector('#rpos-dialog[open] [data-rpos-chat]'); };
    var all = function (sel: string): HTMLElement[] { return Array.prototype.slice.call(document.querySelectorAll(sel)); };

    // the map from the server: person id => [state ("on" | "away" | "seen"), the words]
    var apply = function (people: RposPresenceMap | undefined) {
        map = people || {};
        all('[data-rpos-presence]').forEach(function (el) {
            var e = map[el.getAttribute('data-rpos-presence')!];
            el.classList.toggle('is-online', !!e && e[0] === 'on');
        });
        all('[data-rpos-presence-text]').forEach(function (el) {
            var e = map[el.getAttribute('data-rpos-presence-text')!];
            var text = e ? e[1] : (el.getAttribute('data-rpos-presence-none') || '');
            if (el.textContent !== text) { el.textContent = text; }
            el.hidden = text === '';
            el.classList.toggle('is-online', !!e && e[0] === 'on');
        });
        all('[data-rpos-presence-count]').forEach(function (el) {
            var n = 0;
            (el.getAttribute('data-members') || '').split(',').forEach(function (id) { if (map[id] && map[id][0] === 'on') { n++; } });
            var text = (el.getAttribute('data-total') || '') + (n > 0 ? ' · ' + (el.getAttribute('data-online') || '%1').replace('%1', String(n)) : '');
            if (el.textContent !== text) { el.textContent = text; }
        });
        document.dispatchEvent(new CustomEvent('rpos:presence', { detail: map }));
    };

    var send = function (want: boolean) {
        if (busy) { return; }
        busy = true;
        if (p!.beat) { mark(Date.now()); }
        var body = new FormData();
        if (want) { body.append('want', '1'); }
        fetch(p!.url, { method: 'POST', body: body, credentials: 'same-origin', keepalive: true, priority: 'low', headers: { 'X-CSRF-Token': csrf(), 'HX-Request': 'true' } })
            .then(function (r) {
                // signed out, or the page's token is no longer this sign-in's (signed in again elsewhere): this page stops
                if (r.status === 401 || r.status === 403) { stopped = true; }
                return want && r.status === 200 ? r.json() : null;
            })
            .then(function (json: { people?: RposPresenceMap } | null) { if (json && json.people && chatOpen()) { apply(json.people); } })
            .catch(function () { /* the next beat */ })
            .then(function () { busy = false; });
    };

    var tick = function () {
        if (document.hidden || stopped) { return; }
        var now = Date.now();
        var open = chatOpen();
        if (open && !wasOpen) {
            // the chat was just drawn with what is true now: the next look in POLL
            lastPoll = now;
            if (p!.beat && now - stamp() >= EVERY) { send(false); }
        } else if (open && now - lastPoll >= POLL) {
            lastPoll = now;
            send(true);
        } else if (!open && p!.beat && now - stamp() >= EVERY) {
            send(false);
        }
        wasOpen = open;
    };

    window.rposPresence = { get: function (id) { return map[id] || null; } };

    setInterval(tick, 5000);
    document.addEventListener('visibilitychange', tick);
    window.addEventListener('pageshow', function (e) { if (e.persisted) { tick(); } });
    tick();
})();
