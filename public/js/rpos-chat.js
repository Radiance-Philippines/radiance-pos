/*
 * The live notices and the staff chat in the page (#31, #32), on the events rpos-live.js dispatches:
 * - "notice": the Notice badge takes the server's number; a new notice shows a toast that opens the board; an open
 *   board and the Home page's notices panel load again;
 * - "chat": the Chat badge; the open conversation gets the new messages (the server marks them read), the list its
 *   numbers; with the chat closed, a toast that opens that conversation;
 * - "badge": a read on another tab or device, the numbers only.
 * And the Chat dialog itself: one pane after the other on a phone, Enter sends (Shift+Enter: a new line), messages
 * sent one after another in order however fast they are typed, the view kept at the bottom while the person is there.
 */
(function () {
    'use strict';
    var meta = document.querySelector('meta[name="rpos-live"]');
    var cfg = {};
    try { cfg = JSON.parse((meta && meta.getAttribute('content')) || '{}') || {}; } catch (e) { cfg = {}; }
    var labels = cfg.labels || {};
    var me = parseInt(cfg.me, 10) || 0;
    var pendingThread = null;
    var deferredFetch = false;

    var $ = function (sel, root) { return (root || document).querySelector(sel); };
    var dialog = function () { return document.getElementById('rpos-dialog'); };
    var chat = function () { var d = dialog(); return d && d.open ? $('[data-rpos-chat]', d) : null; };
    var pane = function () { return $('#rpos-chat-messages'); };
    var toast = function (message, type, open) { document.dispatchEvent(new CustomEvent('rpos-toast', { detail: { message: message, type: type, open: open } })); };
    var csrf = function () { var m = $('meta[name="csrf-token"]'); return m ? m.getAttribute('content') : ''; };

    var badges = function (b) {
        if (!b || !window.rposLive) { return; }
        if (b.notice !== undefined) { window.rposLive.badge('[data-rpos-badge="notice"]', b.notice); }
        if (b.chat !== undefined) { window.rposLive.badge('[data-rpos-badge="chat"]', b.chat); }
    };

    // a response's own numbers (HX-Trigger rpos-badges): htmx dispatches them, a fetch() reads its header here
    document.addEventListener('rpos-badges', function (e) { badges(e.detail); });
    var headerBadges = function (r) {
        try { badges((JSON.parse(r.headers.get('HX-Trigger') || '{}') || {})['rpos-badges']); } catch (e) {}
    };

    // ---------------------------------------------------------------- the dialog's shape
    var shape = function () {
        var d = dialog();
        if (!d) { return; }
        var c = $('[data-rpos-chat]', d);
        d.classList.toggle('rpos-dialog-chat', !!c);
        if (c && pendingThread) {
            var id = pendingThread;
            pendingThread = null;
            openThread('t' + id);
        }
    };

    var openThread = function (key) {
        var c = chat();
        if (!c || !window.htmx) { return; }
        htmx.ajax('GET', c.getAttribute('data-open-base') + key, { target: '#rpos-chat-thread', swap: 'innerHTML' });
    };

    var nearBottom = function (el) { return el.scrollHeight - el.scrollTop - el.clientHeight < 90; };
    var toBottom = function (el) { if (el) { el.scrollTop = el.scrollHeight; } };

    // after any change: one copy of each message, one day line per day, the name only above a run, the newest id
    var tidy = function (el) {
        if (!el) { return; }
        var seen = {};
        var day = '';
        var by = '';
        var last = parseInt(el.getAttribute('data-last'), 10) || 0;
        Array.prototype.slice.call(el.children).forEach(function (node) {
            if (node.classList.contains('rpos-chat-day')) {
                var d = node.getAttribute('data-day');
                if (d === day) { node.remove(); return; }
                day = d;
                by = '';
                return;
            }
            if (!node.classList.contains('rpos-chat-msg')) { return; }
            var id = node.getAttribute('data-id');
            if (seen[id]) { node.remove(); return; }
            seen[id] = true;
            if (node.getAttribute('data-day') !== day) {
                day = node.getAttribute('data-day');
                by = '';
            }
            node.classList.toggle('is-cont', node.getAttribute('data-by') === by);
            by = node.getAttribute('data-by');
            last = Math.max(last, parseInt(id, 10) || 0);
        });
        el.setAttribute('data-last', String(last));
        var after = $('[data-rpos-chat-after]');
        if (after) { after.value = String(last); }
        if (Object.keys(seen).length) {
            var empty = $('[data-rpos-chat-empty]', el);
            if (empty) { empty.remove(); }
        }
    };

    var append = function (el, html, force) {
        if (!el || !html) { return; }
        var stick = force || nearBottom(el);
        var box = document.createElement('div');
        box.innerHTML = html;
        Array.prototype.slice.call(box.children).forEach(function (n) {
            if (n.classList.contains('rpos-chat-msg')) { n.classList.add('is-new'); }
            el.appendChild(n);
        });
        if (window.htmx) { htmx.process(el); }
        tidy(el);
        if (stick) { toBottom(el); }
    };

    var fetchNew = function () {
        var el = pane();
        if (!el) { return; }
        if (document.hidden) { deferredFetch = true; return; }
        fetch(el.getAttribute('data-messages') + '?after=' + (el.getAttribute('data-last') || '0'), { headers: { 'HX-Request': 'true' }, credentials: 'same-origin' })
            .then(function (r) { if (!r.ok) { return ''; } headerBadges(r); return r.text(); })
            .then(function (html) { append(pane(), html, false); })
            .catch(function () {});
    };

    var refreshList = (function () {
        var timer = null;
        return function () {
            clearTimeout(timer);
            timer = setTimeout(function () {
                var c = chat();
                var side = $('#rpos-chat-side');
                if (!c || !side || !window.htmx) { return; }
                var open = pane() ? pane().getAttribute('data-key') : '';
                htmx.ajax('GET', c.getAttribute('data-list') + (open ? '?open=' + encodeURIComponent(open) : ''), { target: '#rpos-chat-side', swap: 'innerHTML' });
            }, 250);
        };
    })();

    // ---------------------------------------------------------------- sending, in order
    var queue = Promise.resolve();
    var send = function (form) {
        var box = $('[data-rpos-chat-body]', form);
        var text = box ? box.value : '';
        if (!text.trim()) { return; }
        box.value = '';
        grow(box);
        var url = form.getAttribute('action');
        queue = queue.then(function () {
            var el = pane();
            var body = new URLSearchParams();
            body.set('body', text);
            body.set('after', el ? (el.getAttribute('data-last') || '0') : '0');
            return fetch(url, { method: 'POST', body: body, credentials: 'same-origin', headers: { 'X-CSRF-Token': csrf(), 'HX-Request': 'true', 'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8' } })
                .then(function (r) {
                    if (r.status === 204) { return ''; }
                    if (!r.ok) {
                        var trig = r.headers.get('HX-Trigger');
                        var msg = '';
                        try { msg = (JSON.parse(trig || '{}')['rpos-toast'] || {}).message || ''; } catch (e) { msg = ''; }
                        toast(msg || (dialog() && dialog().getAttribute('data-error-label')) || 'Error', 'danger');
                        if (box && !box.value) { box.value = text; grow(box); }
                        return '';
                    }
                    return r.text();
                })
                .then(function (html) { if (html && pane() && url.indexOf('/' + pane().getAttribute('data-thread')) > -1) { append(pane(), html, true); } })
                .catch(function () {
                    toast((dialog() && dialog().getAttribute('data-error-label')) || 'Error', 'danger');
                    if (box && !box.value) { box.value = text; grow(box); }
                });
        });
    };

    var grow = function (box) {
        if (!box) { return; }
        box.style.height = 'auto';
        box.style.height = Math.min(box.scrollHeight + 2, 140) + 'px';
    };

    document.addEventListener('submit', function (e) {
        var form = e.target.closest && e.target.closest('[data-rpos-chat-compose]');
        if (!form) { return; }
        e.preventDefault();
        send(form);
    });
    document.addEventListener('keydown', function (e) {
        var box = e.target.closest && e.target.closest('[data-rpos-chat-body]');
        if (!box || e.key !== 'Enter' || e.shiftKey || e.isComposing) { return; }
        // a phone keyboard's Enter makes a new line; the send button sends
        if (window.matchMedia('(pointer: coarse)').matches) { return; }
        e.preventDefault();
        e.stopPropagation();
        send(box.form);
    }, true);
    document.addEventListener('input', function (e) {
        if (e.target.matches && e.target.matches('[data-rpos-chat-body]')) { grow(e.target); }
    });

    // ---------------------------------------------------------------- the panes
    document.addEventListener('change', function (e) {
        if (!e.target.matches || !e.target.matches('[data-rpos-chat-new]') || !e.target.value) { return; }
        openThread('d' + e.target.value);
        e.target.value = '';
    });
    document.addEventListener('click', function (e) {
        var back = e.target.closest && e.target.closest('[data-rpos-chat-back]');
        if (back) {
            var c = chat();
            if (c) { c.classList.remove('is-thread'); }
            refreshList();
        }
    });
    document.addEventListener('htmx:afterSettle', function (e) {
        var target = e.detail && e.detail.target;
        if (!target) { return; }
        if (target.id === 'rpos-dialog-message') { shape(); }
        if (target.id === 'rpos-chat-thread') {
            var c = chat();
            if (c) { c.classList.add('is-thread'); }
            var el = pane();
            tidy(el);
            toBottom(el);
            var key = el ? el.getAttribute('data-key') : '';
            document.querySelectorAll('[data-rpos-chat-open]').forEach(function (b) {
                b.classList.toggle('is-open', b.getAttribute('data-rpos-chat-open') === key);
                if (b.getAttribute('data-rpos-chat-open') === key) { b.classList.remove('has-unread'); var u = $('.rpos-chat-unread', b); if (u) { u.remove(); } }
            });
            if (!window.matchMedia('(pointer: coarse)').matches) { var box = $('[data-rpos-chat-body]'); if (box) { box.focus(); } }
        }
        if (target.classList && target.classList.contains('rpos-chat-messages')) { tidy(target); }
        if (target.closest && target.closest('#rpos-chat-messages')) { tidy(pane()); }
    });
    document.addEventListener('htmx:afterSwap', function (e) {
        // the earlier page went in where its button was: keep the same message in view
        var t = e.detail && e.detail.requestConfig && e.detail.requestConfig.elt;
        if (t && t.classList && t.classList.contains('rpos-chat-earlier')) { tidy(pane()); }
    });
    var d0 = dialog();
    if (d0) { d0.addEventListener('close', function () { d0.classList.remove('rpos-dialog-chat'); }); }

    document.addEventListener('visibilitychange', function () {
        if (!document.hidden && deferredFetch) { deferredFetch = false; fetchNew(); }
    });

    // ---------------------------------------------------------------- live events
    document.addEventListener('rpos:live:chat', function (e) {
        var data = e.detail.data || {};
        badges(data.badge);
        var el = pane();
        if (chat()) {
            if (el && String(data.thread_id) === el.getAttribute('data-thread')) { fetchNew(); }
            refreshList();
            return;
        }
        if (parseInt(data.from, 10) === me || document.hidden) { return; }
        var who = (data.name || '') + (data.kind === 'location' && data.branch ? ' · ' + data.branch : '');
        toast(who + ': ' + (data.body || ''), 'info', function () {
            pendingThread = data.thread_id;
            var link = $('.rpos-chat-link');
            if (link) { link.click(); }
        });
    });

    document.addEventListener('rpos:live:badge', function (e) {
        badges((e.detail.data || {}).badge);
        if (chat()) { refreshList(); }
    });

    document.addEventListener('rpos:live:notice', function (e) {
        var data = e.detail.data || {};
        badges(data.badge);
        var list = $('#notice_list');
        if (list && window.htmx && cfg.notice_list) {
            var q = $('#notice_search');
            var cat = $('#category_filter');
            htmx.ajax('GET', cfg.notice_list + '?search=' + encodeURIComponent(q ? q.value : '') + '&category=' + encodeURIComponent(cat ? cat.value : ''), { target: '#notice_list', swap: 'innerHTML' });
        }
        var panel = $('.rpos-home-panel-notices');
        if (panel && window.htmx && cfg.notice_panel) {
            htmx.ajax('GET', cfg.notice_panel, { target: panel, swap: 'innerHTML' });
        }
        if (data.new && !list && !document.hidden && labels.notice) {
            toast(labels.notice.replace('%1', data.title || ''), 'info', '.rpos-notice-link');
        }
    });
})();
